<?php

namespace Tests\Feature\Agent\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Una tienda con la IA atendiendo por WhatsApp, para probar que avisa de un pedido cuando quedó de avisar (0.87.0). */
trait OrderCheckFixtures
{
    use TeamQuestionFixtures;

    public Site $shop;

    /** @var array<string, mixed>|null lo que contesta la tienda por el pedido: `[]` si no responde y null si no existe */
    public ?array $store = null;

    /** Cuántas veces se le preguntó a la tienda. */
    public int $looks = 0;

    /** @param array<string, mixed> $settings */
    public function setUpOrderChecks(array $settings = []): void
    {
        $this->travelTo(now()->setTimezone('America/Bogota')->setDate(2026, 12, 22)->setTime(10, 0)); // un martes a media mañana
        $this->setUpTeamQuestions($settings);
        [$this->shop] = $this->connectedSite($this->ws);
        $this->storeSays('processing', 'En preparación');
        Http::fake(['tienda.co/*' => function (HttpRequest $request) {
            $this->looks++;
            if ($this->store === []) {
                throw new ConnectionException('cURL error 28');
            }

            return $this->store === null ? Http::response(['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'No existe']], 404) : Http::response(['ok' => true, 'data' => $this->store]);
        }]);
    }

    /** @param list<array<string, mixed>> $tracking */
    public function storeSays(string $status, string $label, array $tracking = []): void
    {
        $this->store = ['status' => $status, 'status_label' => $label, 'total' => '282000.00', 'currency' => 'COP', 'created_at' => '2026-12-20T10:00:00Z'] + ($tracking !== [] ? ['tracking' => $tracking] : []);
    }

    /** El cliente pregunta por su pedido y la IA queda de avisarle. */
    public function promise(string $waitingFor = 'shipment', string $reply = 'Todavía no ha salido: está en preparación. Te aviso por aquí apenas salga.', string $number = '10683'): OrderCheck
    {
        FakeAiGateway::install()->callTool('get_order_status', ['order_number' => $number])->callTool('check_later', ['order_number' => $number, 'waiting_for' => $waitingFor])->reply($reply);
        $this->says("¿Ya salió mi pedido {$number}?");

        return $this->check();
    }

    public function check(): OrderCheck
    {
        return ($this->in)(fn () => OrderCheck::query()->orderByDesc('id')->firstOrFail());
    }

    /** El plugin manda el pedido al hub. */
    public function hubOrder(string $status, bool $paid = true, string $number = '10683', ?string $external = null): Order
    {
        return ($this->in)(function () use ($status, $paid, $number, $external) {
            $order = Order::query()->firstOrNew(['site_id' => $this->shop->id, 'external_id' => $external ?? $number]);
            $order->forceFill(['workspace_id' => $this->ws->id, 'number' => $number, 'contact_id' => $this->contact->id, 'status' => $status, 'currency' => 'COP', 'total' => '282000.00',
                'total_ws' => '282000.00', 'is_paid' => $paid, 'created_at' => $order->created_at ?? now()->subDays(2), 'updated_at' => now(), 'projected_at' => now()])->save();

            return $order;
        });
    }

    /** El plugin manda la guía: el envío queda en esa etapa. */
    public function ships(string $stage = 'shipped', string $number = '10683', string $guide = 'SV123456'): OrderShipment
    {
        return ($this->in)(function () use ($stage, $number, $guide) {
            $order = Order::query()->where('number', $number)->first();
            $shipment = OrderShipment::query()->firstOrNew(['site_id' => $this->shop->id, 'order_external_id' => $order->external_id ?? $number]);
            $shipment->forceFill(['workspace_id' => $this->ws->id, 'order_id' => $order?->id, 'order_number' => $number, 'contact_id' => $this->contact->id, 'carrier' => 'Servientrega',
                'tracking_number' => $guide, 'tracking_key' => $guide, 'status' => $stage, 'source' => 'store', 'last_event_at' => now(), 'updated_at' => now()])->save();

            return $shipment;
        });
    }

    /** Pasan unos minutos y corre la revisión de las promesas, como cada 10 minutos. */
    public function review(int $minutes = 10): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('igr:agent:order-checks')->assertSuccessful();
    }

    /** Un flujo de envíos que le escribió a la persona. */
    public function flowTold(string $stage, string $text, string $status = 'completed', string $number = '10683'): FlowRun
    {
        return ($this->in)(function () use ($stage, $text, $status, $number) {
            $run = FlowRun::query()->create(['workspace_id' => $this->ws->id, 'flow_id' => (string) Str::ulid(), 'flow_version_id' => (string) Str::ulid(), 'contact_id' => $this->contact->id,
                'status' => $status, 'next_run_at' => $status === 'completed' ? null : now()->addMinutes(20), 'started_at' => now(),
                'context' => ['trigger' => 'shipment.status_changed', 'props' => ['order_id' => $number, 'number' => $number, 'status' => $stage]]]);
            if ($text !== '') {
                (new Message)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->chat()->channel_account_id, 'channel' => 'whatsapp',
                    'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'utility', 'source_type' => 'flow', 'flow_id' => $run->flow_id, 'idempotency_key' => 'run:'.$run->id.':enviar:1',
                    'status' => 'delivered', 'payload' => ['type' => 'text', 'text' => $text], 'created_at' => now()])->save();
            }

            return $run;
        });
    }

    /** @return list<string> lo que quedó en la historia del chat, de ese tipo */
    public function history(string $kind): array
    {
        return ($this->in)(fn () => array_values(ConversationEvent::query()->where('kind', $kind)->orderBy('id')->get()->map(fn (ConversationEvent $e) => (string) json_encode($e->data))->all()));
    }
}
