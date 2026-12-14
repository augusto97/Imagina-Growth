<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Attribution;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * La nota privada en el pedido de WooCommerce cuando la venta vino de un mensaje (0.45.0): «Venta atribuida a Imagina
 * Growth: automatización “Carrito abandonado” por WhatsApp». Así el dueño ve el resultado en su propia tienda. Va por el
 * comando firmado `order.add_note` (api-connector.md §6), una sola vez por pedido (`ws:{id}:ordernote:{pedido}`), y
 * nunca le llega al cliente. Sin sitio activo o si el sitio no responde, no pasa nada más que el registro (y hasta dos
 * reintentos).
 */
final class NoteAttributedOrder implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public int $uniqueFor = 3600;

    /** Lo que dura la marca de «ya se anotó». */
    private const NOTED_DAYS = 90;

    public function __construct(public string $workspaceIdValue, public string $orderId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SendSiteCommand $command, Branding $branding): void
    {
        $order = Order::query()->find($this->orderId);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $message = $order?->attributed_message_id !== null ? Message::query()->find($order->attributed_message_id) : null;
        $site = $order !== null ? Site::query()->find($order->site_id) : null;
        // Solo a un sitio activo que informó la versión de su plugin (canje o latido): uno que nunca la dijo no se sabe si responde.
        if ($order === null || $workspace === null || $message === null || $site === null || ! $site->isActive()
            || blank($site->plugin_version) || ! ctype_digit((string) $order->external_id)) {
            return;
        }
        $key = self::key($workspace->id, $order->id);
        if (Cache::has($key)) {
            return;
        }
        try {
            $command->handle($site, 'order.add_note', [
                'order_id' => (string) $order->external_id,
                'note' => self::text($branding->for($workspace)->name, $message),
                'customer_note' => false,
            ], timeout: 10);
            Cache::put($key, 1, now()->addDays(self::NOTED_DAYS));
        } catch (RuntimeException $e) {
            Log::info('igr.attribution.order_note_failed', ['workspace' => $workspace->id, 'order' => $order->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 600);
            }
        }
    }

    /** El texto de la nota: de dónde vino la venta, en palabras. */
    public static function text(string $brand, Message $message): string
    {
        $channel = self::channel($message->channel->value);
        $flow = $message->flow_id !== null ? Flow::query()->find($message->flow_id) : null;
        if ($flow !== null) {
            return __('Venta atribuida a :brand: automatización «:name» por :channel.', ['brand' => $brand, 'name' => $flow->name, 'channel' => $channel]);
        }
        $campaign = $message->campaign_id !== null ? Campaign::query()->find($message->campaign_id) : null;
        if ($campaign !== null) {
            return __('Venta atribuida a :brand: campaña «:name» por :channel.', ['brand' => $brand, 'name' => $campaign->name, 'channel' => $channel]);
        }
        if ($message->source_type === 'inbox') {
            return __('Venta atribuida a :brand: enlace enviado en el chat por :channel.', ['brand' => $brand, 'channel' => $channel]);
        }

        return __('Venta atribuida a :brand: mensaje por :channel.', ['brand' => $brand, 'channel' => $channel]);
    }

    public static function key(string $workspaceId, string $orderId): string
    {
        return "ws:{$workspaceId}:ordernote:{$orderId}";
    }

    private static function channel(string $channel): string
    {
        return match ($channel) {
            'whatsapp' => 'WhatsApp',
            'email' => __('correo'),
            'sms' => 'SMS',
            'messenger' => 'Messenger',
            'instagram' => 'Instagram',
            'web' => __('el chat de la web'),
            default => $channel,
        };
    }
}
