<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Jobs;

use App\Domain\Commerce\Models\Order;
use App\Domain\Measurement\Attribution\OrderAttributor;
use App\Domain\Messaging\Attribution\MessageAttributor;
use App\Domain\Messaging\Attribution\NoteAttributedOrder;
use App\Domain\Onsite\Attribution\WidgetAttributor;
use App\Domain\Recommendations\Attribution\OnsiteCommerceAttributor;
use App\Domain\Referrals\Attribution\ReferralAttributor;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * AttributeOrder (hub/CLAUDE.md §9) al llegar un order.paid en vivo: canales (paso 1), mensaje (paso 2, con la nota en el
 * pedido de WooCommerce), referido o afiliado
 * (paso 3), widget (paso 4) y la recomendación o el banner que tocó (paso 5).
 */
final class AttributeOrder implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  array{first_touch?: array<string, mixed>|null, last_touch?: array<string, mixed>|null, anonymous_id?: string|null}  $hints
     */
    public function __construct(public string $workspaceIdValue, public string $siteId, public string $externalOrderId, public array $hints = []) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(OrderAttributor $attributor, MessageAttributor $messages, ReferralAttributor $referrals): void
    {
        $order = Order::query()->where('site_id', $this->siteId)->where('external_id', $this->externalOrderId)->first();
        if ($order === null) {
            return;
        }
        $workspace = Workspace::query()->findOrFail($this->workspaceIdValue);
        $attributor->attribute($workspace, $order, $this->hints);
        // Paso 2: el mensaje (flujo o campaña) que trajo el pedido, y la nota en el pedido de WooCommerce (0.45.0).
        if ($messages->attribute($workspace, $order) !== null) {
            NoteAttributedOrder::dispatch($workspace->id, $order->id)->afterCommit();
        }
        // Paso 3: el cupón o el enlace (?ref=) de un afiliado o de un cliente que refiere (M14).
        $referrals->attribute($workspace, $order, $this->hints);
        // Paso 4: el widget que capturó al contacto en los 7 días anteriores (M12).
        app(WidgetAttributor::class)->attribute($workspace, $order);
        // Paso 5: la recomendación o el banner de la tienda que tocó antes de comprar (W5, 0.30.0).
        app(OnsiteCommerceAttributor::class)->attribute($workspace, $order, $this->hints);
    }
}
