<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Console;

use App\Domain\Commerce\Actions\RequestOrderAction;
use App\Domain\Commerce\Actions\RunOrderAction;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Lo que vence en los pedidos desde el chat (0.48.0), cada 5 minutos: las preguntas sin respuesta en `ASK_HOURS` quedan
 * `expired` y el pago anticipado con el enlace vencido vuelve a contraentrega en la tienda (`RunOrderAction::revert`).
 */
final class OrderActionsCommand extends Command
{
    private const TASK = 'orders.actions';

    protected $signature = 'igr:orders:actions {--limit=300}';

    protected $description = 'Vence las preguntas de pedidos sin respuesta y revierte el pago anticipado sin pagar';

    public function handle(CurrentWorkspace $current, RunOrderAction $run): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $due = OrderAction::withoutWorkspaceScope()->whereIn('status', ['asked', 'link_sent'])
            ->where('expires_at', '<=', now())->orderBy('expires_at')->limit($limit)->get();
        $expired = 0;
        $reverted = 0;
        // Un pedido o un negocio con un dato dañado no deja sin vencer los demás (0.84.0).
        KeepGoing::each(self::TASK, $due->groupBy('workspace_id'), function ($actions) use ($current, $run, &$expired, &$reverted): void {
            $workspace = Workspace::query()->find($actions->first()?->workspace_id);
            if ($workspace === null) {
                return;
            }
            $current->run($workspace, function () use ($actions, $run, &$expired, &$reverted): void {
                KeepGoing::each(self::TASK, $actions, function (OrderAction $action) use ($run, &$expired, &$reverted): void {
                    if ($action->status === 'link_sent') {
                        $reverted += $run->revert($action) === 'reverted' ? 1 : 0;

                        return;
                    }
                    $updated = OrderAction::query()->whereKey($action->id)->where('status', 'asked')->update(['status' => 'expired', 'payload' => null]);
                    if ($updated === 0) {
                        return;
                    }
                    $expired++;
                    $action->status = 'expired';
                    $conversation = $action->conversation_id !== null ? Conversation::query()->find($action->conversation_id) : null;
                    $order = Order::query()->find($action->order_id);
                    if ($conversation !== null && $order !== null) {
                        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'order_action', 'system', RequestOrderAction::eventData($action, RequestOrderAction::number($order)));
                        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'order_action', $conversation->assignee_id));
                    }
                }, fn (OrderAction $action): array => ['workspace' => $action->workspace_id, 'order_action' => $action->id]);
            });
        }, fn ($actions): array => ['workspace' => $actions->first()?->workspace_id]);
        $this->info("expired={$expired} reverted={$reverted}");

        return self::SUCCESS;
    }
}
