<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Actions\HandOverOrderCheck;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderCheckTimes;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderState;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * Le pregunta a la tienda cómo va un pedido del que el agente quedó de avisar (0.87.0, cola `default`), por si el plugin no alcanzó a
 * mandar el cambio al hub: a las 2, a las 8 y a las 20 horas de la promesa. Con novedad, la guarda y la cuenta la siguiente revisión
 * (los flujos de la tienda van primero). Sin novedad en la última, la persona se entera y el chat pasa al equipo
 * (`HandOverOrderCheck::noNews`).
 */
final class LookAtOrder implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1; // si se cae, la revisión lo manda otra vez

    public int $timeout = 60;

    /** Si se pierde, en cuántos minutos lo manda otra vez la revisión. */
    public const RETRY_MINUTES = 30;

    private const LOOKUP_TIMEOUT = 8;

    public function __construct(public string $workspaceIdValue, public string $checkId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SendSiteCommand $command, HandOverOrderCheck $hand): void
    {
        $check = OrderCheck::query()->find($this->checkId);
        if ($check === null || $check->status !== 'pending') {
            return;
        }
        $workspace = Workspace::query()->findOrFail($check->workspace_id);
        $contact = $check->contact_id !== null ? Contact::query()->find($check->contact_id) : null;
        $now = null;
        try {
            $now = $this->ask($command, $workspace, $check, (string) $contact?->phone);
        } catch (SiteCommandRejected $e) {
            if ($e->errorCode === 'not_found') {
                // La tienda ya no lo encuentra con ese teléfono: lo revisa una persona.
                $this->found($check, OrderNews::GONE, new OrderState($check->order_number, 'trash', '', false));

                return;
            }
        } catch (RuntimeException) {
            // No contestó: no se sabe cómo va.
        } catch (Throwable $e) {
            report($e); // contestó algo que no se entiende: cuenta como un intento, para no quedarse preguntando siempre
        }
        $kind = $now?->news($check->waiting_for, $check->seen);
        if ($now !== null && $kind !== null) {
            $this->found($check, $kind, $now);

            return;
        }
        $done = $check->attempts + 1;
        if ($done <= OrderCheckTimes::LAST) {
            $window = Conversation::query()->whereKey($check->conversation_id)->first(['id', 'window_expires_at'])?->window_expires_at;
            $check->forceFill(['attempts' => $done, 'next_at' => OrderCheckTimes::look($done, $check->created_at, $window, FollowUpPlan::timezone($workspace, $contact))])->save();

            return;
        }
        // La última: de noche espera a la mañana, y con el chat ocupado, a la siguiente revisión.
        if (! OrderCheckTimes::isDay(now(), FollowUpPlan::timezone($workspace, $contact)) || $hand->noNews($check, $now) === 'busy') {
            $check->forceFill(['next_at' => now()->addMinutes(5)])->save();
        }
    }

    /** @throws RuntimeException si la tienda no contestó */
    private function ask(SendSiteCommand $command, Workspace $workspace, OrderCheck $check, string $phone): OrderState
    {
        $site = Site::query()->find($check->site_id);
        if ($site === null || $phone === '') {
            throw new RuntimeException('No hay con qué preguntarle a la tienda.');
        }
        $data = $command->handle($site, 'order.status', ['number' => $check->order_number, 'phone' => $phone], timeout: self::LOOKUP_TIMEOUT);
        $order = $check->order_id !== null ? Order::query()->find($check->order_id) : OrderChecks::hubOrder($site->id, $check->contact_id, $check->order_number);

        return OrderState::fromStore($workspace, $site, $check->order_number, $data, $order, ShipmentFacts::forOrderNumber($workspace->id, $site->id, $check->order_number));
    }

    private function found(OrderCheck $check, string $kind, OrderState $order): void
    {
        OrderCheck::query()->whereKey($check->id)->where('status', 'pending')
            ->update(['news' => json_encode(['kind' => $kind, 'order' => $order->toArray(), 'at' => now()->toIso8601String()], JSON_THROW_ON_ERROR), 'attempts' => $check->attempts + 1, 'next_at' => null]);
    }
}
