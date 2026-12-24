<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\Jobs\LookAtOrder;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellOrderNews;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderCheckTimes;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Cada 10 minutos (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): los pedidos de los que el agente quedó de avisar. Mira primero lo
 * que el plugin ya mandó al hub, en lote; con novedad, y de día donde vive la persona, se la cuenta (`TellOrderNews`). Sin novedad, le
 * pregunta a la tienda a las 2, a las 8 y a las 20 horas (`LookAtOrder`).
 */
final class OrderChecksCommand extends Command
{
    protected $signature = 'igr:agent:order-checks';

    protected $description = 'Avisa a los clientes la novedad del pedido que la IA quedó de contarles';

    private const BATCH = 500;

    public function handle(CurrentWorkspace $current): int
    {
        $done = ['told' => 0, 'looked' => 0];
        OrderCheck::withoutWorkspaceScope()->where('status', 'pending')->chunkById(self::BATCH, function (Collection $rows) use ($current, &$done): void {
            foreach ($rows->groupBy('workspace_id') as $workspaceId => $checks) {
                $workspace = Workspace::query()->find($workspaceId);
                if ($workspace === null) {
                    continue;
                }
                try {
                    $current->run($workspace, function () use ($workspace, $checks, &$done): void {
                        $this->workspace($workspace, $checks, $done);
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
        $this->line('Pedidos por avisar: '.json_encode($done));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, OrderCheck>  $checks
     * @param  array{told: int, looked: int}  $done
     */
    private function workspace(Workspace $workspace, Collection $checks, array &$done): void
    {
        $news = OrderChecks::newsOf($workspace, $checks);
        $contacts = $news === [] ? collect() : Contact::query()->whereKey($checks->whereIn('id', array_keys($news))->pluck('contact_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $chats = [];
        foreach ($checks as $check) {
            $ready = $news[$check->id] ?? null;
            if ($ready === null) {
                $done['looked'] += $this->look($workspace, $check) ? 1 : 0;
            } elseif (! isset($chats[$check->conversation_id]) && $this->canTell($workspace, $check, $ready, $contacts->get($check->contact_id))) {
                // Uno por chat: el trabajo cuenta juntas todas las que estén listas.
                $chats[$check->conversation_id] = true;
                OrderCheck::query()->whereKey($check->id)->update(['telling_at' => now()]);
                TellOrderNews::dispatch($workspace->id, $check->id);
                $done['told']++;
            }
        }
    }

    /** De día, con unos minutos para que un flujo de la tienda avise primero y sin otro trabajo contándola ya. */
    private function canTell(Workspace $workspace, OrderCheck $check, OrderNews $news, ?Contact $contact): bool
    {
        return $news->at->lessThanOrEqualTo(now()->subMinutes(OrderChecks::GRACE_MINUTES))
            && ($check->telling_at === null || $check->telling_at->lessThanOrEqualTo(now()->subMinutes(TellOrderNews::BUSY_MINUTES)))
            && OrderCheckTimes::isDay(CarbonImmutable::now(), FollowUpPlan::timezone($workspace, $contact))
            && ! OrderChecks::flowWillTell($news);
    }

    private function look(Workspace $workspace, OrderCheck $check): bool
    {
        if ($check->next_at === null || $check->next_at->isFuture()) {
            return false;
        }
        // Reclamada en una sola escritura: dos revisiones a la vez no le preguntan dos veces a la tienda.
        $mine = OrderCheck::query()->whereKey($check->id)->where('status', 'pending')->where('next_at', $check->next_at)->update(['next_at' => now()->addMinutes(LookAtOrder::RETRY_MINUTES)]);
        if ($mine === 1) {
            LookAtOrder::dispatch($workspace->id, $check->id);
        }

        return $mine === 1;
    }
}
